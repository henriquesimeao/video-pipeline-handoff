<?php

declare(strict_types=1);

use App\Filament\Resources\Animations\AnimationResource;
use App\Filament\Resources\Channels\ChannelResource;
use App\Filament\Resources\Characters\CharacterResource;
use App\Filament\Resources\ProviderPrices\ProviderPriceResource;
use App\Filament\Resources\Templates\TemplateResource;
use App\Filament\Resources\Voices\VoiceResource;
use App\Models\User;
use Filament\Resources\Resource;

dataset('catalog resources', [
    'Canais' => [ChannelResource::class, 'Canais'],
    'Vozes' => [VoiceResource::class, 'Vozes'],
    'Personagens' => [CharacterResource::class, 'Personagens'],
    'Templates' => [TemplateResource::class, 'Templates'],
    'Animações' => [AnimationResource::class, 'Animações'],
    'Preços' => [ProviderPriceResource::class, 'Preços'],
]);

/**
 * @param  class-string<resource>  $resource
 */
it('groups the resource under "Cadastros" with a pt_BR label', function (string $resource, string $label): void {
    expect($resource::getNavigationGroup())->toBe('Cadastros')
        ->and($resource::getNavigationLabel())->toBe($label);
})->with('catalog resources');

/**
 * @param  class-string<resource>  $resource
 */
it('renders the list and create pages', function (string $resource, string $label): void {
    $this->actingAs(User::factory()->create());

    $this->get($resource::getUrl('index'))->assertOk()->assertSee($label)->assertSee('Cadastros');
    $this->get($resource::getUrl('create'))->assertOk();
})->with('catalog resources');

/**
 * @param  class-string<resource>  $resource
 */
it('is not available to guests', function (string $resource): void {
    $this->get($resource::getUrl('index'))->assertRedirect('/admin/login');
})->with('catalog resources');
