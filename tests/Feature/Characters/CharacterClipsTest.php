<?php

declare(strict_types=1);

use App\Domain\Characters\CharacterClipException;
use App\Domain\Characters\CharacterClips;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererServerError;
use App\Enums\AssetType;
use App\Enums\CharacterClipSource;
use App\Models\Asset;
use App\Models\Character;
use App\Models\CharacterClip;
use App\Models\Video;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\ClipFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    ClipFakes::fakeProbe();
});

afterEach(function (): void {
    ClipFakes::removeFolders();
});

function t18aClips(): CharacterClips
{
    return app(CharacterClips::class);
}

/**
 * A video file on the local filesystem (outside the faked disk), like an upload or a folder file.
 */
function t18aVideoFile(string $bytes = 'fake-mp4-bytes', string $name = 'clip.mp4'): string
{
    $directory = ClipFakes::folder([$name => $bytes]);

    return "{$directory}/{$name}";
}

describe('adding clips (decision 104)', function (): void {
    it('stages the file, probes it through the renderer and stores it with the probed facts', function (): void {
        ClipFakes::fakeProbe(fn (): mixed => Http::response(ClipFakes::probe(8_042, 241, 29.97, 1376, 768)));
        $character = Character::factory()->reference()->create();

        $clip = t18aClips()->add($character, t18aVideoFile(), 'C03 aponta.MP4', ['g1', 'E1', 'G1'], 'C03 aponta');

        $probe = ClipFakes::probeRequests();
        expect($clip->wasRecentlyCreated)->toBeTrue()
            ->and($clip->path)->toMatch('#^characters/'.$character->getKey().'/clips/[0-9a-z]{26}\.mp4$#')
            ->and(Storage::disk('local')->get($clip->path))->toBe('fake-mp4-bytes')
            ->and($clip->sha256)->toBe(hash('sha256', 'fake-mp4-bytes'))
            ->and($clip->duration_ms)->toBe(8_042)
            ->and($clip->frames)->toBe(241)
            ->and($clip->fps)->toBe('29.970')
            ->and($clip->width)->toBe(1376)
            ->and($clip->height)->toBe(768)
            ->and($clip->codes)->toBe(['G1', 'E1'])
            ->and($clip->label)->toBe('C03 aponta')
            ->and($clip->reusable)->toBeTrue()
            ->and($clip->source)->toBe(CharacterClipSource::Upload)
            ->and($clip->meta)->toMatchArray(['codec' => 'h264', 'pix_fmt' => 'yuv420p', 'has_audio' => false, 'bytes' => 14])
            ->and($probe)->toHaveCount(1)
            ->and($probe[0]['path'])->toStartWith('characters/'.$character->getKey().'/clips-staging/')
            ->and($probe[0]->header(RendererClient::TOKEN_HEADER))->toBe([RenderFakes::TOKEN])
            // The staged copy was moved into place: nothing is left in staging.
            ->and(Storage::disk('local')->allFiles('characters/'.$character->getKey().'/clips-staging'))->toBe([]);
    });

    it('returns the existing clip for the same bytes, without probing or writing again', function (): void {
        $character = Character::factory()->reference()->create();
        $first = t18aClips()->add($character, t18aVideoFile('same'), 'a.mp4');
        $second = t18aClips()->add($character, t18aVideoFile('same'), 'b.webm', ['E1'], 'outro');

        expect($second->getKey())->toBe($first->getKey())
            ->and($second->wasRecentlyCreated)->toBeFalse()
            ->and(CharacterClip::query()->count())->toBe(1)
            ->and(ClipFakes::probeRequests())->toHaveCount(1)
            ->and(Storage::disk('local')->allFiles('characters/'.$character->getKey().'/clips'))->toBe([$first->path]);
    });

    it('accepts the same bytes in another character', function (): void {
        $a = t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile('same'), 'a.mp4');
        $b = t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile('same'), 'a.mp4');

        expect($b->getKey())->not->toBe($a->getKey());
    });

    it('refuses codes the character does not have, before writing anything', function (): void {
        $character = Character::factory()->reference()->create();

        expect(fn () => t18aClips()->add($character, t18aVideoFile(), 'a.mp4', ['E1', 'x9', 'Z1']))
            ->toThrow(CharacterClipException::class, 'Código(s) que o personagem não tem: X9, Z1. Códigos do personagem: E1, E2, G1.');

        expect(CharacterClip::query()->count())->toBe(0)
            ->and(ClipFakes::probeRequests())->toBe([])
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('refuses other formats, empty files and a sprites character', function (string $name, string $bytes, bool $sprites, string $message): void {
        $character = $sprites ? Character::factory()->create() : Character::factory()->reference()->create();

        expect(fn () => t18aClips()->add($character, t18aVideoFile($bytes, $name), $name))->toThrow(CharacterClipException::class, $message);
        expect(Storage::disk('local')->allFiles())->toBe([]);
    })->with([
        'gif' => ['clip.gif', 'x', false, '«clip.gif» não é um vídeo MP4, MOV ou WebM.'],
        'empty' => ['clip.mp4', '', false, 'O arquivo está vazio.'],
        'sprites' => ['clip.mp4', 'x', true, 'Só personagens por referências têm banco de clipes.'],
    ]);

    it('refuses a file above 500 MB', function (): void {
        $path = t18aVideoFile('x');
        $handle = fopen($path, 'r+');
        ftruncate($handle, CharacterClips::MAX_BYTES + 1);
        fclose($handle);

        expect(fn () => t18aClips()->add(Character::factory()->reference()->create(), $path, 'big.mp4'))
            ->toThrow(CharacterClipException::class, 'O clipe tem 500,0 MB; o máximo é 500 MB.');
    });

    it('refuses a file without a video stream (422 invalid_media) and removes the staged copy', function (): void {
        ClipFakes::fakeProbe(fn (): mixed => Http::response(['error' => ['code' => 'invalid_media', 'message' => 'no video stream']], 422));
        $character = Character::factory()->reference()->create();

        expect(fn () => t18aClips()->add($character, t18aVideoFile(), 'audio-only.mp4'))
            ->toThrow(CharacterClipException::class, 'O arquivo não tem vídeo legível');

        expect(CharacterClip::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('says the renderer is unreachable when the probe fails otherwise', function (): void {
        ClipFakes::fakeProbe(fn (): mixed => Http::response(['error' => ['code' => 'probe_failed', 'message' => 'ffprobe crashed']], 500));

        expect(fn () => t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile(), 'a.mp4'))
            ->toThrow(CharacterClipException::class, 'Não foi possível ler o clipe no renderer');
        expect(Storage::disk('local')->allFiles())->toBe([])
            ->and(ClipFakes::probeRequests())->toHaveCount(1);
    });

    it('waits the Retry-After and asks again when the probe slots are busy (T18h)', function (): void {
        Sleep::fake();
        ClipFakes::fakeProbe(fn (Request $request, int $number): mixed => $number <= 2
            ? Http::response(['error' => ['code' => 'busy', 'message' => 'all probe slots taken']], 503, ['Retry-After' => $number === 1 ? '1' : '3'])
            : Http::response(ClipFakes::probe()));

        $clip = t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile(), 'a.mp4');

        expect($clip->frames)->toBe(192)
            ->and(ClipFakes::probeRequests())->toHaveCount(3);
        Sleep::assertSleptTimes(2);
        Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(3)->seconds()]);
    });

    it('caps the wait and gives a clear error after 3 retries (T18h)', function (): void {
        Sleep::fake();
        ClipFakes::fakeProbe(fn (): mixed => Http::response(['error' => ['code' => 'busy', 'message' => 'all probe slots taken']], 503, ['Retry-After' => '600']));

        expect(fn () => t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile(), 'a.mp4'))
            ->toThrow(CharacterClipException::class, 'O renderer está ocupado lendo outros vídeos');

        expect(ClipFakes::probeRequests())->toHaveCount(4)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
        Sleep::assertSleptTimes(3);
        Sleep::assertSequence([Sleep::for(10)->seconds(), Sleep::for(10)->seconds(), Sleep::for(10)->seconds()]);
    });

    it('does not retry a probe that is refused for another reason (T18h)', function (): void {
        Sleep::fake();
        ClipFakes::fakeProbe(fn (): mixed => Http::response(['error' => ['code' => 'engine_unavailable', 'message' => 'down']], 503));

        expect(fn () => t18aClips()->add(Character::factory()->reference()->create(), t18aVideoFile(), 'a.mp4'))
            ->toThrow(CharacterClipException::class, 'Não foi possível ler o clipe no renderer');

        expect(ClipFakes::probeRequests())->toHaveCount(1);
        Sleep::assertNeverSlept();
    });
});

describe('probe client', function (): void {
    it('reads the /probe answer and refuses an incomplete one', function (): void {
        ClipFakes::fakeProbe(fn (Request $request, int $number): mixed => Http::response($number === 1 ? ClipFakes::probe() : ['duration_ms' => 1_000]));
        $client = app(RendererClient::class);

        $probe = $client->probe('characters/x/clips/.staging/a.mp4');

        expect($probe->durationMs)->toBe(8_000)
            ->and($probe->frames)->toBe(192)
            ->and($probe->fps)->toBe(24.0)
            ->and($probe->codec)->toBe('h264')
            ->and($probe->hasAudio)->toBeFalse()
            ->and(fn () => $client->probe('characters/x/clips/.staging/a.mp4'))->toThrow(RendererServerError::class, 'invalid_response')
            ->and(fn () => $client->probe('../etc/passwd'))->toThrow(InvalidArgumentException::class);
    });
});

describe('changing and deleting clips', function (): void {
    it('updates codes, label and «Reutilizável», validating the codes', function (): void {
        $character = Character::factory()->reference()->create();
        $clip = ClipFakes::clip($character);

        t18aClips()->update($clip, ['e2', 'G1'], '  aponta  ', false);

        expect($clip->refresh()->codes)->toBe(['E2', 'G1'])
            ->and($clip->label)->toBe('aponta')
            ->and($clip->reusable)->toBeFalse()
            ->and(fn () => t18aClips()->update($clip, ['Q1'], null, true))->toThrow(CharacterClipException::class);
    });

    it('deletes the row and the file when nothing else uses it', function (): void {
        $clip = ClipFakes::clip(Character::factory()->reference()->create());

        t18aClips()->delete($clip);

        expect($clip->fresh())->toBeNull()
            ->and(Storage::disk('local')->exists($clip->path))->toBeFalse();
    });

    it('keeps the file while a video asset points to it', function (): void {
        $clip = ClipFakes::clip(Character::factory()->reference()->create());
        Asset::factory()->create([
            'video_id' => Video::factory(),
            'type' => AssetType::Visual,
            'scene_key' => 's001',
            'disk' => 'local',
            'path' => $clip->path,
            'meta' => ['kind' => 'clip', 'clip_id' => $clip->getKey()],
        ]);

        t18aClips()->delete($clip);

        expect($clip->fresh())->toBeNull()
            ->and(Storage::disk('local')->exists($clip->path))->toBeTrue();
    });
});
