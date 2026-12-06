<?php

declare(strict_types=1);

use App\Enums\AnimationFormat;
use App\Enums\VideoStatus;
use App\Filament\Resources\Animations\AnimationResource;
use App\Filament\Resources\Animations\Pages\CreateAnimation;
use App\Filament\Resources\Animations\Pages\EditAnimation;
use App\Filament\Resources\Animations\Pages\ListAnimations;
use App\Filament\Resources\Animations\Pages\ViewAnimation;
use App\Http\Controllers\AnimationMediaController;
use App\Models\Animation;
use App\Models\Channel;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AnimationFakes;

beforeEach(function (): void {
    Storage::fake('local');
    $this->actingAs(User::factory()->create());
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function animationForm(array $overrides = []): array
{
    return [
        'name' => 'Engrenagens',
        'key' => 'gears',
        'channel_id' => null,
        'file' => AnimationFakes::upload('gears.json', AnimationFakes::json(['fr' => 24, 'op' => 48])),
        'loopable' => true,
        'license' => 'Lottie Simple License',
        'source_url' => 'https://lottiefiles.com/gears',
        ...$overrides,
    ];
}

/**
 * First validation message of an animation form field after trying to create it.
 *
 * @param  array<string, mixed>  $data
 */
function animationCreateError(array $data, string $field): ?string
{
    return Livewire::test(CreateAnimation::class)
        ->fillForm(animationForm($data))
        ->call('create')
        ->assertHasFormErrors([$field])
        ->errors()
        ->first("data.{$field}");
}

/**
 * An animation row with its file on the faked disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function storedAnimation(array $attributes = []): Animation
{
    $json = AnimationFakes::json();
    $animation = Animation::factory()->create([
        'key' => 'gears',
        'sha256' => hash('sha256', $json),
        'size_bytes' => strlen($json),
        ...$attributes,
    ]);
    Storage::disk('local')->put($animation->path, $json);

    return $animation;
}

describe('navigation', function (): void {
    it('is in the Cadastros group with a pt_BR label', function (): void {
        expect(AnimationResource::getNavigationGroup())->toBe('Cadastros')
            ->and(AnimationResource::getNavigationLabel())->toBe('Animações');
    });

    it('renders the list, create and view pages for the signed-in user', function (): void {
        $animation = storedAnimation();

        $this->get(AnimationResource::getUrl('index'))->assertOk()->assertSee('Animações');
        $this->get(AnimationResource::getUrl('create'))->assertOk();
        $this->get(AnimationResource::getUrl('view', ['record' => $animation]))->assertOk()->assertSee('Baixar o arquivo');
        $this->get(AnimationResource::getUrl('edit', ['record' => $animation]))->assertOk();
    });

    it('is not available to guests', function (): void {
        auth()->logout();

        $this->get(AnimationResource::getUrl('index'))->assertRedirect('/admin/login');
    });
});

describe('list', function (): void {
    it('shows the key, scope, length and file of each animation', function (): void {
        $channel = Channel::factory()->create(['name' => 'Science Daily']);
        $global = storedAnimation(['key' => 'gears', 'frames' => 60, 'fps' => '30.000', 'size_bytes' => 2_048]);
        $own = storedAnimation(['key' => 'pulley', 'channel_id' => $channel->getKey(), 'format' => AnimationFormat::Lottie, 'frames' => 45, 'fps' => '29.970', 'size_bytes' => 3_145_728]);

        Livewire::test(ListAnimations::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$global, $own])
            ->assertTableColumnStateSet('scope', 'Global', $global)
            ->assertTableColumnStateSet('scope', 'Science Daily', $own)
            ->assertTableColumnStateSet('duration', '2,00 s (60 quadros a 30 qps)', $global)
            ->assertTableColumnStateSet('duration', '1,50 s (45 quadros a 29,97 qps)', $own)
            ->assertTableColumnFormattedStateSet('size_bytes', 'Lottie JSON · 2,0 KB', $global)
            ->assertTableColumnFormattedStateSet('size_bytes', 'dotLottie · 3,0 MB', $own)
            ->assertTableColumnFormattedStateSet('loopable', 'Não', $global);
    });

    it('lets the key be copied', function (): void {
        $animation = storedAnimation();

        Livewire::test(ListAnimations::class)
            ->assertTableColumnExists('key', fn ($column): bool => $column->isCopyable($column->getState()), $animation);
    });

    it('filters by scope and by format', function (): void {
        $channel = Channel::factory()->create();
        $global = storedAnimation(['key' => 'a']);
        $own = storedAnimation(['key' => 'b', 'channel_id' => $channel->getKey(), 'format' => AnimationFormat::Lottie]);
        $other = storedAnimation(['key' => 'c', 'channel_id' => Channel::factory()->create()->getKey()]);

        Livewire::test(ListAnimations::class)
            ->filterTable('scope', 'global')
            ->assertCanSeeTableRecords([$global])
            ->assertCanNotSeeTableRecords([$own, $other])
            ->filterTable('scope', $channel->getKey())
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$global, $other])
            ->removeTableFilter('scope')
            ->filterTable('format', 'lottie')
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$global, $other]);
    });

    it('labels the channel of the animation when it was deleted', function (): void {
        $channel = Channel::factory()->create(['name' => 'Old Channel']);
        $animation = storedAnimation(['channel_id' => $channel->getKey()]);
        $channel->delete();

        Livewire::test(ListAnimations::class)
            ->assertTableColumnStateSet('scope', 'Old Channel (excluído)', $animation);
    });
});

describe('create', function (): void {
    it('uploads a Lottie JSON and reads its properties from the file', function (): void {
        Livewire::test(CreateAnimation::class)
            ->fillForm(animationForm(['tags' => ['gear', 'machine']]))
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $animation = Animation::query()->sole();

        expect($animation->key)->toBe('gears')
            ->and($animation->name)->toBe('Engrenagens')
            ->and($animation->channel_id)->toBeNull()
            ->and($animation->format)->toBe(AnimationFormat::Json)
            ->and($animation->frames)->toBe(48)
            ->and($animation->fps)->toBe('24.000')
            ->and($animation->width)->toBe(512)
            ->and($animation->loopable)->toBeTrue()
            ->and($animation->license)->toBe('Lottie Simple License')
            ->and($animation->source_url)->toBe('https://lottiefiles.com/gears')
            ->and($animation->tags)->toBe(['gear', 'machine'])
            ->and(Storage::disk('local')->exists($animation->path))->toBeTrue()
            ->and($animation->path)->toMatch("#^animations/{$animation->getKey()}-[0-9a-z]{8}\\.json$#");
    });

    it('uploads a dotLottie for a channel', function (): void {
        $channel = Channel::factory()->create();

        Livewire::test(CreateAnimation::class)
            ->fillForm(animationForm([
                'key' => 'pulley',
                'channel_id' => $channel->getKey(),
                'file' => AnimationFakes::upload('pulley.lottie', (string) file_get_contents(AnimationFakes::dotLottie(['op' => 90]))),
                'license' => null,
                'source_url' => null,
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $animation = Animation::query()->sole();

        expect($animation->channel_id)->toBe($channel->getKey())
            ->and($animation->format)->toBe(AnimationFormat::Lottie)
            ->and($animation->frames)->toBe(90)
            ->and($animation->path)->toEndWith('.lottie');
    });

    it('requires the file', function (): void {
        Livewire::test(CreateAnimation::class)
            ->fillForm(animationForm(['file' => null]))
            ->call('create')
            ->assertHasFormErrors(['file' => 'required']);

        expect(Animation::withTrashed()->count())->toBe(0);
    });

    it('shows a file that is not an acceptable animation as an error on the upload field', function (string $contents, string $message): void {
        expect(animationCreateError(['file' => AnimationFakes::upload('bad.json', $contents)], 'file'))->toContain($message);

        expect(Animation::withTrashed()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([]);
    })->with([
        'not JSON' => ['<svg/>', 'não é uma animação Lottie válida'],
        'no frames' => [AnimationFakes::json(['op' => 0]), '«ip» e «op»'],
        'an expression' => [AnimationFakes::json(['layers' => [['ks' => ['x' => 'time']]]]), 'expressões'],
        'an external image' => [AnimationFakes::json(['assets' => [['id' => 'i', 'u' => 'images/', 'p' => 'a.png', 'e' => 0]]]), 'arquivo externo'],
    ]);

    it('removes the temporary upload when the file is refused, and when it is accepted', function (): void {
        animationCreateError(['file' => AnimationFakes::upload('bad.json', 'not an animation')], 'file');

        expect(Storage::disk('local')->allFiles('livewire-tmp'))->toBe([]);

        Livewire::test(CreateAnimation::class)
            ->fillForm(animationForm())
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Storage::disk('local')->allFiles('livewire-tmp'))->toBe([]);
    });

    it('refuses a dotLottie with two animations on the upload field', function (): void {
        $path = AnimationFakes::dotLottie(manifest: ['animations' => [['id' => 'a'], ['id' => 'b']]]);

        expect(animationCreateError(['file' => AnimationFakes::upload('two.lottie', (string) file_get_contents($path))], 'file'))
            ->toContain('mais de uma animação');
    });

    it('validates the key, the name and the link', function (array $data, string $field): void {
        animationCreateError($data, $field);
    })->with([
        'key is required' => [['key' => ''], 'key'],
        'key has capital letters' => [['key' => 'Gears'], 'key'],
        'key has dashes' => [['key' => 'my-gears'], 'key'],
        'key is too long' => [['key' => str_repeat('a', 65)], 'key'],
        'name is required' => [['name' => ''], 'name'],
        'link is not a URL' => [['source_url' => 'not a url'], 'source_url'],
    ]);

    it('rejects a second global with the same key and points to a deleted one', function (): void {
        $first = storedAnimation(['key' => 'gears']);

        expect(animationCreateError([], 'key'))->toBe('Já existe uma animação global com esta chave.');

        $first->delete();

        expect(animationCreateError([], 'key'))->toBe('Já existe uma animação global excluída com esta chave — restaure-a na lista de excluídas.');
    });

    it('allows the same key in a channel and among the globals, but not twice in a channel', function (): void {
        $channel = Channel::factory()->create();
        storedAnimation(['key' => 'gears']);

        Livewire::test(CreateAnimation::class)
            ->fillForm(animationForm(['channel_id' => $channel->getKey()]))
            ->call('create')
            ->assertHasNoFormErrors();

        expect(animationCreateError(['channel_id' => $channel->getKey()], 'key'))->toBe('Este canal já tem uma animação com esta chave.');
    });
});

describe('edit', function (): void {
    it('changes the metadata without a file, keeping the file and its properties', function (): void {
        $animation = storedAnimation(['name' => 'Old', 'loopable' => false]);
        $sha = $animation->sha256;

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm(['name' => 'New', 'loopable' => true, 'license' => 'CC0', 'tags' => ['one']])
            ->call('save')
            ->assertHasNoFormErrors();

        $animation->refresh();

        expect($animation->name)->toBe('New')
            ->and($animation->loopable)->toBeTrue()
            ->and($animation->license)->toBe('CC0')
            ->and($animation->tags)->toBe(['one'])
            ->and($animation->sha256)->toBe($sha)
            ->and(Storage::disk('local')->exists($animation->path))->toBeTrue();
    });

    it('replaces the file and re-reads its properties', function (): void {
        $animation = storedAnimation();
        $json = AnimationFakes::json(['fr' => 60, 'op' => 180, 'w' => 200, 'h' => 100]);

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm(['file' => AnimationFakes::upload('new.json', $json)])
            ->call('save')
            ->assertHasNoFormErrors();

        $animation->refresh();

        expect($animation->frames)->toBe(180)
            ->and($animation->fps)->toBe('60.000')
            ->and($animation->width)->toBe(200)
            ->and($animation->sha256)->toBe(hash('sha256', $json))
            ->and(Storage::disk('local')->get($animation->path))->toBe($json);
    });

    it('keeps the animation when the new file is refused', function (): void {
        $animation = storedAnimation();
        $sha = $animation->sha256;

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm(['name' => 'Changed', 'file' => AnimationFakes::upload('bad.json', 'not an animation')])
            ->call('save')
            ->assertHasFormErrors(['file']);

        expect($animation->refresh()->sha256)->toBe($sha)
            ->and($animation->name)->not->toBe('Changed')
            ->and(Storage::disk('local')->allFiles('livewire-tmp'))->toBe([]);
    });

    it('moves the animation to a new file path when the file is replaced, removing the old file', function (): void {
        $animation = storedAnimation();
        $old = $animation->path;

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm(['file' => AnimationFakes::upload('new.json', AnimationFakes::json(['op' => 90]))])
            ->call('save')
            ->assertHasNoFormErrors();

        $animation->refresh();

        expect($animation->path)->not->toBe($old)
            ->and($animation->frames)->toBe(90)
            ->and(Storage::disk('local')->exists($old))->toBeFalse()
            ->and(Storage::disk('local')->exists($animation->path))->toBeTrue()
            ->and(Storage::disk('local')->allFiles('livewire-tmp'))->toBe([]);
    });

    it('refuses a new file, a new key or a new channel while an unpublished video uses the animation', function (string $change, string $field): void {
        $animation = storedAnimation();
        AnimationFakes::video('gears', VideoStatus::Approved, 'The brake story');
        $sha = $animation->sha256;
        $path = $animation->path;

        $form = match ($change) {
            'file' => ['file' => AnimationFakes::upload('new.json', AnimationFakes::json(['op' => 90]))],
            'key' => ['key' => 'other'],
            'channel' => ['channel_id' => Channel::factory()->create()->getKey()],
        };

        $component = Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm($form)
            ->call('save')
            ->assertHasFormErrors([$field]);

        expect($component->errors()->first("data.{$field}"))->toContain('«The brake story»');

        $animation->refresh();

        expect($animation->sha256)->toBe($sha)
            ->and($animation->key)->toBe('gears')
            ->and($animation->channel_id)->toBeNull()
            ->and($animation->path)->toBe($path)
            ->and(Storage::disk('local')->allFiles('animations'))->toBe([$path]);
    })->with([
        'file' => ['file', 'file'],
        'key' => ['key', 'key'],
        'channel' => ['channel', 'key'],
    ]);

    it('still edits the metadata of a used animation', function (): void {
        $animation = storedAnimation();
        AnimationFakes::video('gears', VideoStatus::Review);

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->fillForm(['name' => 'Renamed', 'loopable' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($animation->refresh()->name)->toBe('Renamed');
    });

    it('does not count the animation itself when checking the key', function (): void {
        $animation = storedAnimation();

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('refuses a key another animation of the same scope holds', function (): void {
        storedAnimation(['key' => 'gears']);
        $other = storedAnimation(['key' => 'pulley']);

        Livewire::test(EditAnimation::class, ['record' => $other->getRouteKey()])
            ->fillForm(['key' => 'gears'])
            ->call('save')
            ->assertHasFormErrors(['key']);
    });

    it('shows the channel of the animation when it was deleted, and refuses to save it', function (): void {
        $channel = Channel::factory()->create(['name' => 'Old Channel']);
        $animation = storedAnimation(['channel_id' => $channel->getKey()]);
        $channel->delete();

        Livewire::test(EditAnimation::class, ['record' => $animation->getRouteKey()])
            ->assertFormFieldExists('channel_id', fn ($field): bool => ($field->getOptions()[$channel->getKey()] ?? null) === 'Old Channel (excluído)')
            ->call('save')
            ->assertHasFormErrors(['channel_id']);
    });
});

describe('view', function (): void {
    it('shows what was read from the file', function (): void {
        $animation = storedAnimation(['frames' => 90, 'fps' => '30.000', 'width' => 800, 'height' => 600, 'size_bytes' => 4_096]);

        Livewire::test(ViewAnimation::class, ['record' => $animation->getRouteKey()])
            ->assertOk()
            ->assertSee('800×600')
            ->assertSee('3,00 s (90 quadros a 30 qps)')
            ->assertSee('4,0 KB')
            ->assertSee($animation->sha256)
            ->assertSee(AnimationMediaController::url($animation));
    });
});

describe('delete and restore', function (): void {
    it('soft deletes and restores an animation', function (): void {
        $animation = storedAnimation();

        Livewire::test(ListAnimations::class)
            ->callAction(TestAction::make('delete')->table($animation))
            ->assertNotified();

        expect($animation->fresh()?->trashed())->toBeTrue()
            ->and(Storage::disk('local')->exists($animation->path))->toBeTrue();

        Livewire::test(ListAnimations::class)
            ->filterTable('trashed', 'only')
            ->callAction(TestAction::make('restore')->table($animation));

        expect($animation->fresh()?->trashed())->toBeFalse();
    });

    it('refuses to delete while a video in production uses it, with the reason', function (): void {
        $animation = storedAnimation();
        AnimationFakes::video('gears', VideoStatus::Producing, 'The brake story');

        Livewire::test(ListAnimations::class)
            ->callAction(TestAction::make('delete')->table($animation))
            ->assertNotified('Não foi possível excluir a animação');

        expect($animation->fresh()?->trashed())->toBeFalse();
    });

    it('refuses to delete from the view page too', function (): void {
        $animation = storedAnimation();
        AnimationFakes::video('gears', VideoStatus::Review, 'The brake story');

        Livewire::test(ViewAnimation::class, ['record' => $animation->getRouteKey()])
            ->callAction('delete')
            ->assertNotified('Não foi possível excluir a animação');

        expect($animation->fresh()?->trashed())->toBeFalse();
    });

    it('deletes once the video is published', function (): void {
        $animation = storedAnimation();
        AnimationFakes::video('gears', VideoStatus::Published);

        Livewire::test(ListAnimations::class)->callAction(TestAction::make('delete')->table($animation));

        expect($animation->fresh()?->trashed())->toBeTrue();
    });

    it('does not offer force delete', function (): void {
        $animation = storedAnimation();
        $animation->delete();

        expect(AnimationResource::canForceDelete($animation))->toBeFalse()
            ->and(AnimationResource::canForceDeleteAny())->toBeFalse();
    });
});

describe('download route', function (): void {
    it('sends the file as an attachment named after the key', function (): void {
        $animation = storedAnimation(['key' => 'gears']);

        $response = $this->get(AnimationMediaController::url($animation));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('gears.json')
            ->and(file_get_contents($response->baseResponse->getFile()->getPathname()))->toBe(AnimationFakes::json());
    });

    it('sends a dotLottie as a zip named .lottie', function (): void {
        $animation = Animation::factory()->dotLottie()->create(['key' => 'pulley']);
        Storage::disk('local')->put($animation->path, 'PK-bytes');

        $response = $this->get(AnimationMediaController::url($animation));

        $response->assertOk()->assertHeader('Content-Type', 'application/zip');
        expect($response->headers->get('Content-Disposition'))->toContain('pulley.lottie');
    });

    it('serves a deleted animation too, and answers 404 when the file is gone', function (): void {
        $animation = storedAnimation();
        $animation->delete();

        $this->get(AnimationMediaController::url($animation))->assertOk();

        Storage::disk('local')->delete($animation->path);

        $this->get(AnimationMediaController::url($animation))->assertNotFound();
    });

    it('answers 404 for an unknown animation', function (): void {
        $this->get(route(AnimationMediaController::ROUTE, ['animation' => '019af3c2-7b1c-7d2e-8f3a-000000000000']))->assertNotFound();
    });

    it('requires the panel login', function (): void {
        $animation = storedAnimation();
        auth()->logout();

        $this->get(AnimationMediaController::url($animation))->assertRedirect('/admin/login');
    });
});
